<?php

namespace App\Exceptions\Core;

use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Penolakan penuh bagi pengguna yang semua cabangnya nonaktif atau terhapus (sisa SEC-19). Dibedakan dari
 * `HttpResponseException` biasa supaya handler pengecualian tidak mengganti halaman pemberitahuannya dengan halaman `Error`
 * generik, sedangkan respons 403 lain tetap diganti seperti sebelumnya.
 */
class NoUsableBranchException extends HttpResponseException {}
