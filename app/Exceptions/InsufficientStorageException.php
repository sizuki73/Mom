<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Ruang penyimpanan server habis saat menulis unggahan audio.
 *
 * Berbeda dari galat tulis biasa, kondisi ini tidak akan pulih dengan
 * mengulang bagian yang sama tanpa membebaskan ruang atau menaikkan kuota.
 */
class InsufficientStorageException extends RuntimeException {}
