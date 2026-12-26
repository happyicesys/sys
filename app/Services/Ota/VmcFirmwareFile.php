<?php

namespace App\Services\Ota;

/**
 * A signed VMC firmware file (mark1-apk `./gradlew :app:signVmcFirmware`): the program, its signature, the
 * signature's length (2 bytes, little-endian) and the 8 characters HIVMCSG1. Only the shape is checked here, to
 * catch a wrong or unsigned file at upload; the machine checks the signature itself (VmcImage.java).
 */
final class VmcFirmwareFile
{
    /** 917, the first firmware of our own. The supplier's 916 (0x394) and older cannot update over the cable. */
    public const FIRST_UPDATABLE = 0x395;

    /** From our 1001 (0x1001) on, the hex form is the version's name. */
    private const NAMED_IN_HEX = 0x1000;

    private const TRAILER = 'HIVMCSG1';

    private const MIN_BYTES = 0x10000;

    private const MAX_BYTES = 0x1C800;

    private const VERSION_AT = 0x200;

    private function __construct(public readonly int $version, public readonly int $programBytes) {}

    /**
     * The version as people know it. A VMC reports a plain number, but its blue display and the machine pages show it
     * in hex: 4099 is 0x1003, our "1003". The supplier's versions also went by the plain number, so those carry both:
     * "392 (914)".
     */
    public static function label(int $version): string
    {
        return $version >= self::NAMED_IN_HEX ? dechex($version) : dechex($version)." ({$version})";
    }

    /** The name a new file gets when none is typed: 4099 is "1003", 919 stays "919". */
    public static function name(int $version): string
    {
        return $version >= self::NAMED_IN_HEX ? dechex($version) : (string) $version;
    }

    /** The file's facts, or why it is not one. */
    public static function read(string $bytes): self|string
    {
        if (strlen($bytes) < self::MIN_BYTES) {
            return 'That file is too small to be VMC firmware.';
        }
        if (substr($bytes, -8) !== self::TRAILER) {
            return 'That firmware file is not signed. Sign it first; machines refuse an unsigned file.';
        }
        $size = strlen($bytes) - 10 - unpack('v', substr($bytes, -10, 2))[1];
        if ($size < self::MIN_BYTES || $size > self::MAX_BYTES) {
            return 'That file does not have the size of VMC firmware.';
        }
        ['stack' => $stack, 'start' => $start] = unpack('Vstack/Vstart', $bytes);
        if ($stack >> 16 !== 0x2000 || $start < 0x08010000 || $start >= 0x08010000 + $size) {
            return 'That file is not VMC firmware.';
        }
        $version = unpack('V', substr($bytes, self::VERSION_AT, 4))[1];
        if ($version < self::FIRST_UPDATABLE || $version > 0xFFFF) {
            return 'That firmware is older than 917 and cannot be sent this way.';
        }

        return new self($version, $size);
    }
}
