<?php

return [
    'title'              => 'Kunci Masa Pajak PPN',
    'description'        => 'Dokumen berefek pajak bertanggal pada atau sebelum tanggal kunci tidak dapat dibuat, diubah, atau dibatalkan. Kunci ini terpisah dari penutupan periode akuntansi.',
    'date'               => 'Tanggal kunci',
    'date_help'          => 'Kosongkan untuk tanpa kunci. Isi dengan akhir masa pajak yang sudah dilaporkan (mis. 31 Oktober).',
    'current_none'       => 'Belum ada kunci.',
    'current'            => 'Terkunci sampai :date.',
    'reason'             => 'Alasan',
    'reason_placeholder' => 'Wajib bila tanggal dimundurkan atau kunci dilepas',
    'save'               => 'Simpan kunci',
    'saved'              => 'Kunci masa pajak diperbarui.',
    'unchanged'          => 'Tanggal kunci tidak berubah.',
    'read_only'          => 'Mengubah kunci memerlukan izin kunci masa pajak.',
    'enforcement_off'    => 'Penegakan periode sedang nonaktif, jadi kunci masa pajak belum berlaku. Aktifkan penegakan periode agar kunci berlaku.',
    'history'            => 'Riwayat perubahan',
    'history_empty'      => 'Belum ada perubahan.',
    'history_row'        => ':old menjadi :new oleh :user',
    'none'               => 'tanpa kunci',
    'errors'             => [
        'tax_invoice_locked' => 'Faktur Pajak bertanggal :date berada pada masa pajak yang sudah dikunci (sampai :lock). Geser tanggal kunci lebih dulu bila memang perlu diubah.',
        'journal_locked'     => 'Jurnal berakun PPN bertanggal :date berada pada masa pajak yang sudah dikunci (sampai :lock). Gunakan tanggal sesudah tanggal kunci, atau geser tanggal kunci lebih dulu.',
        'void_locked'        => 'Pembatalan ditolak: jurnal berakun PPN bertanggal :date berada pada masa pajak yang sudah dikunci (sampai :lock). Geser tanggal kunci lebih dulu, atau gunakan dokumen koreksi sesudah tanggal kunci.',
        'future_date'        => 'Tanggal kunci tidak boleh di masa depan.',
        'reason_required'    => 'Alasan wajib diisi saat tanggal kunci dimundurkan atau kunci dilepas.',
    ],
];
