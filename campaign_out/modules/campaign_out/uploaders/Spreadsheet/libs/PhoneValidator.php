<?php

class PhoneValidator
{
    private static $validDdds = array(
        11, 12, 13, 14, 15, 16, 17, 18, 19,
        21, 22, 24, 27, 28,
        31, 32, 33, 34, 35, 37, 38,
        41, 42, 43, 44, 45, 46, 47, 48, 49,
        51, 53, 54, 55,
        61, 62, 63, 64, 65, 66, 67, 68, 69,
        71, 73, 74, 75, 77, 79,
        81, 82, 83, 84, 85, 86, 87, 88, 89,
        91, 92, 93, 94, 95, 96, 97, 98, 99,
    );

    public static function normalize($raw)
    {
        $digits = preg_replace('/\D+/', '', (string)$raw);
        if (strlen($digits) > 11 && substr($digits, 0, 2) === '55') {
            $digits = substr($digits, 2);
        }
        return $digits;
    }

    public static function isValid($raw)
    {
        $digits = self::normalize($raw);
        if ($digits === '') {
            return false;
        }
        if ($digits[0] === '0') {
            $len = strlen($digits);
            if ($len !== 11 && $len !== 12) {
                return false;
            }
            return self::isValidLocalNumber(substr($digits, 1));
        }
        return self::isValidLocalNumber($digits);
    }

    private static function isValidLocalNumber($digits)
    {
        $len = strlen($digits);
        if ($len < 10 || $len > 11) {
            return false;
        }
        if (preg_match('/^(\d)\1+$/', $digits)) {
            return false;
        }
        $ddd = (int)substr($digits, 0, 2);
        if (!in_array($ddd, self::$validDdds, true)) {
            return false;
        }
        if ($len === 11 && $digits[2] !== '9') {
            return false;
        }
        return true;
    }

    public static function extractDdd($raw)
    {
        $digits = self::normalize($raw);
        if ($digits === '') {
            return null;
        }
        if ($digits[0] === '0') {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) < 10) {
            return null;
        }
        return (int)substr($digits, 0, 2);
    }

    public static function applyOutboundPrefix($raw, $localDdd, $enabled)
    {
        $digits = self::normalize($raw);
        if ($digits === '' || !$enabled) {
            return $digits;
        }
        $localDdd = (int)$localDdd;
        if ($localDdd < 11 || $localDdd > 99) {
            return $digits;
        }
        if ($digits[0] === '0') {
            return $digits;
        }
        $ddd = self::extractDdd($digits);
        if (is_null($ddd) || $ddd === $localDdd) {
            return $digits;
        }
        return '0'.$digits;
    }

    public static function formatForDial($raw, $localDdd = null, $addLdPrefix = false)
    {
        $digits = self::normalize($raw);
        if ($addLdPrefix && !is_null($localDdd)) {
            $digits = self::applyOutboundPrefix($digits, $localDdd, true);
        }
        return self::isValid($digits) ? $digits : null;
    }
}
