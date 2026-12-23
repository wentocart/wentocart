<?php

namespace App\Domain\Security;

use InvalidArgumentException;

/**
 * Minimal CBOR (RFC 8949) decoder for WebAuthn attestation objects and COSE keys.
 *
 * Supports unsigned/negative integers, byte strings (returned as CborBytes), text strings,
 * arrays, maps (int or text keys) and the simple values false/true/null/undefined.
 * Floats, tags, indefinite lengths, byte-string map keys and duplicate keys are refused:
 * CTAP2 authenticators never emit them. Any problem throws InvalidArgumentException.
 */
final class Cbor
{
    private const MAX_DEPTH = 16;

    private function __construct(private readonly string $data, private int $pos = 0) {}

    /**
     * Decode one item starting at $offset; $offset is moved past it.
     */
    public static function decode(string $data, int &$offset = 0): mixed
    {
        if ($offset < 0 || $offset >= strlen($data)) {
            throw new InvalidArgumentException('CBOR: no data.');
        }
        $reader = new self($data, $offset);
        $value = $reader->item(0);
        $offset = $reader->pos;

        return $value;
    }

    /**
     * Decode a buffer that must hold exactly one item.
     */
    public static function decodeAll(string $data): mixed
    {
        $offset = 0;
        $value = self::decode($data, $offset);
        if ($offset !== strlen($data)) {
            throw new InvalidArgumentException('CBOR: trailing bytes.');
        }

        return $value;
    }

    private function item(int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('CBOR: nested too deep.');
        }
        $initial = ord($this->take(1));
        $major = $initial >> 5;
        $info = $initial & 0x1F;

        if ($major === 7) {
            return match ($info) {
                20 => false,
                21 => true,
                22, 23 => null,
                default => throw new InvalidArgumentException('CBOR: unsupported simple value or float.'),
            };
        }
        $arg = $this->argument($info);

        switch ($major) {
            case 0:
                return $arg;
            case 1:
                return -1 - $arg;
            case 2:
                return new CborBytes($this->take($arg));
            case 3:
                $text = $this->take($arg);
                if (! mb_check_encoding($text, 'UTF-8')) {
                    throw new InvalidArgumentException('CBOR: invalid UTF-8 text.');
                }

                return $text;
            case 4:
                $this->guardCount($arg);
                $list = [];
                for ($i = 0; $i < $arg; $i++) {
                    $list[] = $this->item($depth + 1);
                }

                return $list;
            case 5:
                $this->guardCount($arg * 2);
                $map = [];
                for ($i = 0; $i < $arg; $i++) {
                    $key = $this->item($depth + 1);
                    if (! is_int($key) && ! is_string($key)) {
                        throw new InvalidArgumentException('CBOR: unsupported map key.');
                    }
                    // PHP turns numeric strings into int keys; refuse so "3" cannot pose as 3.
                    if (is_string($key) && is_int(array_key_first([$key => true]))) {
                        throw new InvalidArgumentException('CBOR: unsupported map key.');
                    }
                    if (array_key_exists($key, $map)) {
                        throw new InvalidArgumentException('CBOR: duplicate map key.');
                    }
                    $map[$key] = $this->item($depth + 1);
                }

                return $map;
            default:
                throw new InvalidArgumentException('CBOR: tags are not supported.');
        }
    }

    private function argument(int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        $value = match ($info) {
            24 => ord($this->take(1)),
            25 => unpack('n', $this->take(2))[1],
            26 => unpack('N', $this->take(4))[1],
            27 => unpack('J', $this->take(8))[1],
            default => throw new InvalidArgumentException('CBOR: indefinite or reserved length.'),
        };
        if ($value < 0) {
            // 64-bit value above PHP_INT_MAX.
            throw new InvalidArgumentException('CBOR: integer too large.');
        }

        return $value;
    }

    /** Each element needs at least one byte, so a count beyond the remaining bytes is bogus. */
    private function guardCount(int $count): void
    {
        if ($count > strlen($this->data) - $this->pos) {
            throw new InvalidArgumentException('CBOR: truncated.');
        }
    }

    private function take(int $length): string
    {
        if ($length < 0 || $length > strlen($this->data) - $this->pos) {
            throw new InvalidArgumentException('CBOR: truncated.');
        }
        $chunk = substr($this->data, $this->pos, $length);
        $this->pos += $length;

        return $chunk;
    }
}
