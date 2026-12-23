<?php

namespace App\Domain\Security;

/**
 * A CBOR byte string (major type 2), kept apart from text strings so callers can tell them apart.
 */
final class CborBytes
{
    public function __construct(public readonly string $value) {}
}
