<?php

namespace App\Exceptions\Finances;

use Illuminate\Validation\ValidationException;

/**
 * Alokasi pembayaran ditolak (Finance Fase 4, Requirement 5.3, 5.7, 7.7; design.md "Error Handling"): melebihi sisa
 * dokumen atau jumlah pembayaran, pihak berbeda, arah salah, status tidak sah, mata uang tidak didukung, atau isian
 * tidak valid. Turunan `ValidationException` sehingga di jalur HTTP menjadi galat form (422) dan di dalam transaksi
 * persetujuan menggulung seluruh persetujuan. Buat lewat `InvalidAllocationException::withMessages()`.
 */
class InvalidAllocationException extends ValidationException {}
