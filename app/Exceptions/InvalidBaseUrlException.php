<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Base URL provider ditolak karena melanggar aturan alamat tujuan.
 *
 * Galat ini permanen: mencoba lagi tidak akan mengubah hasilnya.
 */
class InvalidBaseUrlException extends RuntimeException {}
