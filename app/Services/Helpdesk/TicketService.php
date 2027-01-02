<?php

namespace App\Services\Helpdesk;

use App\Exceptions\Core\BusinessRuleException;
use App\Models\Core\FormatingSeries;
use App\Models\Helpdesk\Ticket;
use App\Models\Helpdesk\TicketResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TicketService {
    /** @var list<string> Kolom tiket yang tampil di riwayat dan menentukan apakah perubahan dicatat. */
    private const array HISTORY_FIELDS = [
        'assign_to_id',
        'assign_to_type',
        'type',
        'priority',
        'subject',
        'status',
        'progress',
        'start_date',
        'due_date',
        'end_date',
    ];

    /**
     * Pasangan assign_to_id + assign_to_type dari payload form ({id, type}).
     * Dipusatkan di sini agar tidak ada alur yang lupa menulis type saat id di-set.
     *
     * @return array{assign_to_id: ?string, assign_to_type: ?string}
     */
    private function assigneeAttributes(array $data): array {
        $id   = $data['assign_to']['id'] ?? null;
        $type = $data['assign_to']['type'] ?? null;

        return [
            'assign_to_id'   => $id === '' ? null : $id,
            'assign_to_type' => $type === '' ? null : $type,
        ];
    }

    /** Samakan tanggal masukan (termasuk ISO berzona waktu) ke zona aplikasi agar perbandingan perubahan akurat. */
    private function normalizeDate(mixed $value): ?Carbon {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->setTimezone((string) config('app.timezone'));
    }

    /** Cek apakah isi editor punya konten yang tampak (teks non-spasi, gambar, atau garis pemisah). */
    private function hasVisibleContent(mixed $content): bool {
        if (! \is_string($content) || $content === '') {
            return false;
        }
        if (preg_match('/<(?:img|hr)\b/i', $content) === 1) {
            return true;
        }
        $text = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return (preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $text) ?? '') !== '';
    }

    /** @param  array<string, mixed>  $data  @return array<string, mixed> */
    private function normalizeComparableFields(array $data): array {
        if (array_key_exists('progress', $data) && $data['progress'] !== null && $data['progress'] !== '') {
            $data['progress'] = (int) $data['progress'];
        }
        foreach (['start_date', 'due_date', 'end_date'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $this->normalizeDate($data[$field]);
            }
        }

        return $data;
    }

    public function create(array $data): Ticket {
        $data['code']          = FormatingSeries::generate(Ticket::class, $data);
        $data['created_by_id'] = Auth::id();
        $data                  = [...$data, ...$this->assigneeAttributes($data)];
        $data['start_date'] ??= now();
        $data = $this->completeWhenDone($data);

        $ticket = Ticket::create(Arr::except($data, ['content', 'content_json']));

        TicketResponse::create([
            'ticket_id'      => $ticket->id,
            'user_id'        => Auth::id(),
            'assign_to_id'   => $ticket->assign_to_id,
            'assign_to_type' => $ticket->assign_to_type,
            'type'           => $ticket->type,
            'priority'       => $ticket->priority,
            'subject'        => $ticket->subject,
            'status'         => $ticket->status,
            'progress'       => $ticket->progress,
            'start_date'     => $ticket->start_date,
            'due_date'       => $ticket->due_date,
            'content'        => $data['content'] ?? null,
            'content_json'   => $data['content_json'] ?? null,
        ]);

        return $ticket;
    }

    public function update(Ticket $ticket, array $data): Ticket {
        $data = $this->normalizeComparableFields(
            Arr::except([...$data, ...$this->assigneeAttributes($data)], ['content', 'content_json']),
        );

        DB::transaction(function () use ($ticket, $data): void {
            $this->lockOpenTicket($ticket);
            $ticket->fillForUpdate($this->completeWhenDone($data, $ticket->end_date));

            // PUT ikut masuk riwayat, hanya bila isian yang tampil di riwayat berubah (keputusan 1 Januari 2027).
            if ($ticket->wasChanged(self::HISTORY_FIELDS)) {
                $this->recordSnapshot($ticket);
            }
        });

        return $ticket;
    }

    /** Riwayat berisi keadaan tiket saat ini, tanpa komentar. */
    private function recordSnapshot(Ticket $ticket): void {
        TicketResponse::create([
            'ticket_id' => $ticket->id,
            'user_id'   => Auth::id(),
            ...$ticket->only(self::HISTORY_FIELDS),
        ]);
    }

    /** Tiket selesai tidak diubah lagi (spec `helpdesk-tiket` 3). */
    private function assertNotDone(Ticket $ticket): void {
        if ($ticket->status->value === 'done') {
            throw new BusinessRuleException(__('helpdesk/ticket.already_done'));
        }
    }

    /**
     * Baris tiket dikunci dan keadaannya disalin dari baris terkunci, supaya kiriman yang bersamaan tidak sama-sama
     * lolos. Panggil di dalam transaksi.
     */
    private function lockOpenTicket(Ticket $ticket): void {
        $locked = Ticket::query()->whereKey($ticket->getKey())->lockForUpdate()->firstOrFail();
        $ticket->setRawAttributes($locked->getAttributes(), true)->unsetRelations();
        $this->assertNotDone($ticket);
    }

    /**
     * Tiket yang menjadi Done selalu berprogres 100 dan punya tanggal selesai.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function completeWhenDone(array $data, mixed $currentEndDate = null): array {
        if (($data['status'] ?? null) !== 'done') {
            return $data;
        }

        return [...$data, 'progress' => 100, 'end_date' => $data['end_date'] ?? $currentEndDate ?? now()];
    }

    public function markDone(Ticket $ticket): Ticket {
        return DB::transaction(function () use ($ticket): Ticket {
            $this->lockOpenTicket($ticket);
            $ticket->update([
                'status'   => 'done',
                'progress' => 100,
                'end_date' => now(),
            ]);
            $this->recordSnapshot($ticket);

            return $ticket;
        });
    }

    public function resolveFromDeploy(Ticket $ticket, string $version): bool {
        $alreadySettled = in_array($ticket->status->value, ['resolved', 'done']);

        if (! $alreadySettled) {
            $ticket->update([
                'status'         => 'resolved',
                'progress'       => 90,
                'end_date'       => now(),
                'assign_to_id'   => $ticket->created_by_id,
                'assign_to_type' => 'user',
            ]);
        }

        TicketResponse::create([
            'ticket_id'      => $ticket->id,
            'user_id'        => null,
            'assign_to_id'   => $ticket->created_by_id,
            'assign_to_type' => 'user',
            'type'           => $ticket->type,
            'priority'       => $ticket->priority,
            'subject'        => $ticket->subject,
            'status'         => 'resolved',
            'progress'       => 90,
            'start_date'     => $ticket->start_date,
            'due_date'       => $ticket->due_date,
            'end_date'       => now(),
            'content'        => "Diselesaikan pada deploy {$version}.",
            'content_json'   => null,
        ]);

        return $alreadySettled;
    }

    public function updateTicket(Ticket $ticket, array $data): ?TicketResponse {
        $assignee = $this->assigneeAttributes($data);

        $attributes = $this->normalizeComparableFields([
            ...$assignee,
            'type'       => $data['type'],
            'priority'   => $data['priority'],
            'subject'    => $data['subject'],
            'status'     => $data['status'],
            'progress'   => $data['progress'],
            'start_date' => $data['start_date'],
            'due_date'   => $data['due_date'] ?? null,
        ]);
        $hasContent = $this->hasVisibleContent($data['content'] ?? null);

        return DB::transaction(function () use ($ticket, $attributes, $data, $hasContent): ?TicketResponse {
            $this->lockOpenTicket($ticket);
            $ticket->fillForUpdate($this->completeWhenDone($attributes, $ticket->end_date));

            // Dialog "Update Ticket" tanpa perubahan nilai dan tanpa komentar tidak membuat riwayat (keputusan 1 Januari 2027).
            if (! $hasContent && ! $ticket->wasChanged(self::HISTORY_FIELDS)) {
                return null;
            }

            return TicketResponse::create([
                'ticket_id' => $ticket->id,
                'user_id'   => Auth::id(),
                ...$ticket->only(self::HISTORY_FIELDS),
                'content'      => $hasContent ? $data['content'] : null,
                'content_json' => $hasContent ? ($data['content_json'] ?? null) : null,
            ]);
        });
    }
}
